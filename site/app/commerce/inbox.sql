-- The existing (market,shop,kind,remote) key and local replies survive the upgrade.
ALTER TABLE cm_thread ADD COLUMN account INTEGER NOT NULL DEFAULT 0;
ALTER TABLE cm_thread ADD COLUMN dialog TEXT NOT NULL DEFAULT '';
ALTER TABLE cm_thread ADD COLUMN direction TEXT NOT NULL DEFAULT '';
ALTER TABLE cm_thread ADD COLUMN head INTEGER NOT NULL DEFAULT 1;
ALTER TABLE cm_thread ADD COLUMN moderation TEXT NOT NULL DEFAULT '';
ALTER TABLE cm_thread ADD COLUMN detail_key TEXT NOT NULL DEFAULT '';
CREATE INDEX cm_inbox_list ON cm_thread(head,state,created DESC,id DESC);
CREATE INDEX cm_chat_history ON cm_thread(shop,account,dialog,created DESC,id DESC) WHERE kind='chat';
CREATE UNIQUE INDEX cm_chat_head ON cm_thread(shop,account,dialog) WHERE kind='chat' AND head=1;

-- Read-only work is deliberately separate from externally visible reply jobs.
CREATE TABLE cm_inbox_fetch (
 thread INTEGER PRIMARY KEY REFERENCES cm_thread ON DELETE CASCADE,
 cursor TEXT NOT NULL DEFAULT '', due INTEGER NOT NULL, error TEXT NOT NULL DEFAULT '');
CREATE INDEX cm_inbox_due ON cm_inbox_fetch(due,thread);
CREATE TABLE cm_inbox_part (
 thread INTEGER NOT NULL REFERENCES cm_thread ON DELETE CASCADE, remote TEXT NOT NULL,
 role TEXT NOT NULL, body TEXT NOT NULL, moderation TEXT NOT NULL, created INTEGER,
 PRIMARY KEY(thread,remote));
-- Pre-3.2 filters and offsets don't apply to the new API requests. Replaying is idempotent.
UPDATE cm_sync SET cursor='' WHERE name LIKE '%.question' OR name LIKE '%.review';
