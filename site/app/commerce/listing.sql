-- Category metadata is scoped by destination and the product type. A refreshed schema invalidates old approvals.
CREATE TABLE cm_category_schema (
 channel TEXT NOT NULL, category INTEGER NOT NULL, type_id INTEGER NOT NULL, fingerprint TEXT NOT NULL,
 fields TEXT NOT NULL, checked INTEGER NOT NULL, PRIMARY KEY(channel,category,type_id)
);
CREATE TABLE cm_dictionary_option (
 channel TEXT NOT NULL, category INTEGER NOT NULL, type_id INTEGER NOT NULL, attribute INTEGER NOT NULL,
 value_id INTEGER NOT NULL, value TEXT NOT NULL, schema_stamp TEXT NOT NULL, checked INTEGER NOT NULL,
 PRIMARY KEY(channel,category,type_id,attribute,value_id)
);
CREATE INDEX cm_dictionary_purge ON cm_dictionary_option(checked);
CREATE TABLE cm_listing (
 id INTEGER PRIMARY KEY, product INTEGER NOT NULL REFERENCES products(id) ON DELETE CASCADE,
 channel TEXT NOT NULL, map_stamp TEXT NOT NULL, stamp TEXT NOT NULL, revision INTEGER NOT NULL,
 data TEXT NOT NULL, actor TEXT NOT NULL, updated INTEGER NOT NULL, UNIQUE(product,channel)
);
CREATE TABLE cm_listing_revision(
 listing INTEGER NOT NULL REFERENCES cm_listing(id) ON DELETE CASCADE, revision INTEGER NOT NULL, data TEXT NOT NULL,
 map_stamp TEXT NOT NULL, stamp TEXT NOT NULL, actor TEXT NOT NULL, created INTEGER NOT NULL, PRIMARY KEY(listing,revision)
);
