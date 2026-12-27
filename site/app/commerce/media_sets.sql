-- Owner-selected, private JPEGs for this product. No writes to storefront photos or draft content.
CREATE TABLE cm_media_bundle (
 product INTEGER PRIMARY KEY REFERENCES products(id) ON DELETE CASCADE,
 draft INTEGER NOT NULL REFERENCES cm_draft(id) ON DELETE CASCADE,
 ticket TEXT NOT NULL UNIQUE, source TEXT NOT NULL, positions TEXT NOT NULL, assets TEXT NOT NULL,
 actor TEXT NOT NULL, updated INTEGER NOT NULL
);
CREATE INDEX cm_media_bundle_draft ON cm_media_bundle(draft);
