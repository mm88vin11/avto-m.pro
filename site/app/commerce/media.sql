-- Original product photography stays intact. Only approved files can get public URLs.
CREATE TABLE cm_media_asset(
 id INTEGER PRIMARY KEY, draft INTEGER NOT NULL REFERENCES cm_draft(id) ON DELETE CASCADE,
 position INTEGER NOT NULL CHECK(position BETWEEN 0 AND 6),
 filename TEXT NOT NULL UNIQUE, digest TEXT NOT NULL, created INTEGER NOT NULL,
 visible INTEGER, UNIQUE(draft,position)
);
CREATE INDEX cm_media_unused ON cm_media_asset(visible,created);
CREATE TABLE cm_publication(
 id INTEGER PRIMARY KEY, product INTEGER NOT NULL REFERENCES products(id) ON DELETE CASCADE,
 market TEXT NOT NULL, shop INTEGER NOT NULL, digest TEXT NOT NULL, actor TEXT NOT NULL,
 task TEXT NOT NULL DEFAULT '', state TEXT NOT NULL, detail TEXT NOT NULL DEFAULT '',
 created INTEGER NOT NULL, updated INTEGER NOT NULL, UNIQUE(market,shop,digest)
);
CREATE INDEX cm_publication_product ON cm_publication(product,id);
